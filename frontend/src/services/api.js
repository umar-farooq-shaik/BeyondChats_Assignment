import axios from 'axios';
import { API_BASE_URL } from '../config';

const api = axios.create({
  baseURL: API_BASE_URL,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  },
});

export const articleService = {
  /**
   * Fetch all articles with pagination
   */
  async getAll(page = 1, perPage = 15) {
    const response = await api.get('/articles', {
      params: { page, per_page: perPage },
    });
    return response.data;
  },

  /**
   * Fetch a single article by ID
   */
  async getById(id) {
    const response = await api.get(`/articles/${id}`);
    return response.data;
  },
};

export default api;

